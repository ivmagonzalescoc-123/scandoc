<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * What the app sends to sign up.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    protected function signUp(array $changes = []): array
    {
        return [
            'first_name' => 'Ana',
            'last_name' => 'Cruz',
            'phone' => '0917 123 4567',
            'email' => 'ana@example.com',
            'password' => 'secret-pass',
            'terms_version' => config('membership.terms_version'),
            'device_name' => 'Pixel',
            ...$changes,
        ];
    }

    /**
     * What the real app says about the phone.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, string>
     */
    protected function phone(string $id = 'a', array $changes = []): array
    {
        return [
            'X-Device-Id' => str_repeat($id, 64),
            'X-Device-Name' => 'Samsung SM-A546E, Android 14',
            'X-App-Version' => '0.2.0',
            'X-App-Signature' => config('membership.app_signatures')[0],
            'X-Premium-Uses' => '0',
            'CF-Connecting-IP' => '112.198.1.1',
            ...$changes,
        ];
    }
}
