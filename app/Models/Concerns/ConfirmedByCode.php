<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Something that waits for a code from an email. Each request has its own
 * token, which only the phone that asked has, so a code only works there.
 */
trait ConfirmedByCode
{
    public const MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: static, 1: string, 2: string} With the token for the phone and the code for the email.
     */
    public static function createWithCode(array $data): array
    {
        $token = Str::random(40);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $waiting = static::create([
            ...$data,
            'token' => self::hashToken($token),
            'code' => self::hashCode($code, $token),
            'expires_at' => now()->addMinutes(self::MINUTES),
        ]);

        return [$waiting, $token, $code];
    }

    /**
     * Finds the request the code belongs to, and counts the try.
     *
     * @throws ValidationException
     */
    public static function findByCode(string $token, string $code): static
    {
        $waiting = static::where('token', self::hashToken($token))->where('expires_at', '>', now())->first();

        // Counted before checking, so guesses sent at the same time all count.
        $counted = $waiting !== null && static::whereKey($waiting->id)
            ->where('attempts', '<', self::MAX_ATTEMPTS)->increment('attempts') === 1;

        if (! $counted) {
            throw self::codeExpired();
        }

        if (! hash_equals($waiting->code, self::hashCode(trim($code), $token))) {
            throw ValidationException::withMessages(['code' => ['That code isn’t right. Check the newest email from ScanDoc.']]);
        }

        return $waiting;
    }

    public static function codeExpired(): ValidationException
    {
        return ValidationException::withMessages(['code' => ['This code no longer works. Ask for a new one.']]);
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * With the app key, so the short codes can't be worked out from the database.
     */
    private static function hashCode(string $code, string $token): string
    {
        return hash_hmac('sha256', "$token|$code", (string) config('app.key'));
    }
}
