<?php

namespace App\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Consistent JSON errors for the mobile API (/api/*):
 *
 *   { "message": "Human readable text", "code": "machine_code", "errors": { "field": ["..."] } }
 *
 * `errors` is present for validation failures only. Internal details (exception class, SQL, stack traces, file paths)
 * are never sent, whatever APP_DEBUG says. Requests outside /api/* are not touched: every callback returns null.
 */
final class ApiExceptionRenderer
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => self::isApi($request) || $request->expectsJson());

        $exceptions->render(function (Throwable $e, Request $request): ?JsonResponse {
            if (! self::isApi($request)) {
                return null;
            }

            return self::toResponse($e);
        });
    }

    public static function isApi(Request $request): bool
    {
        return $request->is('api') || $request->is('api/*');
    }

    private static function toResponse(Throwable $e): JsonResponse
    {
        if ($e instanceof ValidationException) {
            return self::json('validation_failed', $e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        if ($e instanceof AuthenticationException) {
            return self::json('unauthenticated', 'Unauthenticated.', 401);
        }

        if ($e instanceof AuthorizationException) {
            return self::json('forbidden', 'This action is not allowed.', 403);
        }

        if ($e instanceof ModelNotFoundException) {
            return self::json('not_found', 'Not found.', 404);
        }

        if ($e instanceof ThrottleRequestsException) {
            return self::json('too_many_requests', 'Too many requests. Please wait a moment and try again.', 429, [], $e->getHeaders());
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            [$code, $message] = match ($status) {
                400 => ['bad_request', 'Bad request.'],
                401 => ['unauthenticated', 'Unauthenticated.'],
                403 => ['forbidden', 'This action is not allowed.'],
                404 => ['not_found', 'Not found.'],
                405 => ['method_not_allowed', 'Method not allowed.'],
                410 => ['gone', 'This resource is no longer available.'],
                419 => ['session_expired', 'Session expired.'],
                429 => ['too_many_requests', 'Too many requests. Please wait a moment and try again.'],
                503 => ['service_unavailable', 'The service is temporarily unavailable. Please try again shortly.'],
                default => [$status >= 500 ? 'server_error' : 'http_error', $status >= 500 ? 'Something went wrong. Please try again.' : 'Request failed.'],
            };

            return self::json($code, $message, $status, [], $e->getHeaders());
        }

        report($e);

        return self::json('server_error', 'Something went wrong. Please try again.', 500);
    }

    private static function json(string $code, string $message, int $status, array $extra = [], array $headers = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code] + $extra, $status, $headers + ['Cache-Control' => 'no-store']);
    }
}
