<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class ApplicationToken
{
    public const MIN_DELAY_MS = 2000;

    private const LIFETIME_SECONDS = 1800;

    public static function issue(): string
    {
        $payload = now()->getTimestampMs().'.'.Str::random(32);

        return $payload.'.'.self::signature($payload);
    }

    public static function consume(?string $token): bool
    {
        if (! preg_match('/^(\d{13}\.\w{32})\.([a-f0-9]{64})$/D', $token ?? '', $parts)) {
            return false;
        }

        [, $payload, $signature] = $parts;
        if (! hash_equals(self::signature($payload), $signature)) {
            return false;
        }

        $age = now()->getTimestampMs() - (int) substr($payload, 0, 13);
        if ($age < self::MIN_DELAY_MS || $age >= self::LIFETIME_SECONDS * 1000) {
            return false;
        }

        // Не снимаем блокировку до истечения токена, даже при одновременных POST.
        return Cache::lock('application:used:'.$signature, self::LIFETIME_SECONDS)->get();
    }

    private static function signature(string $payload): string
    {
        return hash_hmac('sha256', 'application|'.csrf_token().'|'.$payload, config('app.key'));
    }
}
