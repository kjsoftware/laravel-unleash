<?php

namespace JWebb\Unleash\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes to the channel in unleash.log_channel. Logging runs inside the fallbacks of a feature
 * check, so a logger that fails (an unwritable file, a missing channel) must never turn a flag
 * check into an exception.
 */
final class UnleashLog
{
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        try {
            Log::channel(self::channel())->{$level}($message, $context);
        } catch (Throwable) {
            // Nothing left to report to: the flag check itself has to go on.
        }
    }

    /** An empty UNLEASH_LOG_CHANNEL means the default channel, like an unset one. */
    private static function channel(): ?string
    {
        $channel = config('unleash.log_channel');

        return is_string($channel) && trim($channel) !== '' ? $channel : null;
    }
}
