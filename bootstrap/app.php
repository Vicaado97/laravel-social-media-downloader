<?php

use App\Media\MediaError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware()
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontReport([MediaError::class]);
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*', 'web/*')) {
                return null;
            }

            if ($e instanceof MediaError) {
                return response()->json(['error' => $e->details()], $e->status);
            }

            if ($e instanceof ValidationException) {
                return response()->json(['error' => [
                    'code' => 'VALIDATION_FAILED', 'message' => 'Check the request fields.', 'fields' => $e->errors(),
                ]], 422);
            }

            $status = match (true) {
                $e instanceof AuthenticationException => 401,
                $e instanceof HttpExceptionInterface => $e->getStatusCode(),
                default => 500,
            };
            [$code, $message] = match ($status) {
                401 => ['UNAUTHENTICATED', 'A valid API token is required.'],
                403 => ['FORBIDDEN', 'This action or download link is unavailable.'],
                404 => ['NOT_FOUND', 'Resource not found.'],
                405 => ['METHOD_NOT_ALLOWED', 'Check the HTTP method.'],
                419 => ['SESSION_EXPIRED', 'Your session expired. Refresh this page and try again.'],
                429 => ['RATE_LIMITED', 'Slow down and retry later.'],
                default => ['REQUEST_FAILED', 'The request could not be completed.'],
            };
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            return response()->json(['error' => compact('code', 'message')], $status, $headers);
        });
    })->create();
