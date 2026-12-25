<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * Mobile numbers. People don't have to give one, but a number belongs to one
 * account. It is not used to log in, so the check for that has no unique index:
 * accounts from before the check may share one, and keep it.
 */
class Phone
{
    public const MESSAGES = [
        'phone.regex' => 'Enter a mobile number like 0917 123 4567, or one that starts with + and the country code.',
        'phone.unique' => 'Another account already uses this number.',
    ];

    /**
     * @return list<mixed>
     */
    public static function rules(?User $owner = null): array
    {
        return [
            'bail', 'nullable', 'string',
            // Philippine mobile numbers are 9 and nine more digits. The app checks the length for every country.
            'regex:/^\+(?:639\d{9}|(?!63)[1-9]\d{7,14})$/D',
            Rule::unique('users', 'phone')->ignore($owner),
        ];
    }

    /**
     * Turns "0917 123 4567" into "+639171234567", and nothing into null.
     * Numbers from elsewhere need their country code.
     */
    public static function international(mixed $phone): mixed
    {
        if (! is_string($phone)) {
            return $phone;
        }

        $digits = preg_replace('/[\s().-]+/', '', $phone);

        return $digits === '' ? null : preg_replace(['/^(?:0|63|0063)(9\d{9})$/', '/^00/'], ['+63$1', '+'], $digits);
    }
}
