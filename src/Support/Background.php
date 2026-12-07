<?php

declare(strict_types=1);

namespace DomainSolutions\Support;

/**
 * Run work after the HTTP response has been sent.
 *
 * PHP-FPM's fastcgi_finish_request() releases the browser and keeps the worker
 * alive, which is how registrar syncs can take minutes without the page
 * waiting. Other SAPIs flush the response and continue as well; the client may
 * keep the connection open longer there, but the request still completes.
 */
final class Background
{
    public static function afterResponse(callable $work): void
    {
        @ignore_user_abort(true);
        @set_time_limit(0);

        if (session_status() === PHP_SESSION_ACTIVE) {
            // Release the session lock so the redirected page can be served
            // while this worker keeps running.
            session_write_close();
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @flush();
        }

        try {
            $work();
        } catch (\Throwable $e) {
            Logger::log('error', 'Background task failed', [
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);
        }
    }
}
