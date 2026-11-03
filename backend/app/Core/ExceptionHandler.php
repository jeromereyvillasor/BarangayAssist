<?php

declare(strict_types=1);

namespace App\Core;

use App\Config\Env;
use Throwable;

/**
 * Converts uncaught exceptions into JSON responses. Internal details are
 * written to storage/logs and never sent to the client, unless APP_DEBUG
 * is explicitly enabled on a local machine.
 */
final class ExceptionHandler
{
    public static function register(): void
    {
        set_exception_handler([self::class, 'handle']);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
    }

    public static function handle(Throwable $e): never
    {
        if ($e instanceof HttpException) {
            Response::error($e->getMessage(), $e->status(), $e->errors());
        }

        self::log($e);

        $message = 'An unexpected server error occurred. Please try again later.';
        if (Env::bool('APP_DEBUG') && Env::get('APP_ENV') === 'local') {
            $message .= ' [' . get_class($e) . ': ' . $e->getMessage() . ']';
        }
        Response::error($message, 500);
    }

    private static function log(Throwable $e): void
    {
        $line = sprintf(
            "[%s] %s: %s in %s:%d\n%s\n\n",
            date('Y-m-d H:i:s'),
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $e->getTraceAsString()
        );
        @file_put_contents(BASE_PATH . '/storage/logs/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
