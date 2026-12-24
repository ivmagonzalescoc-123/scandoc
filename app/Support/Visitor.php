<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Where a request comes from. The address is certain; the rest is what the app
 * says about the phone, which a changed app can leave out or make up.
 */
final readonly class Visitor
{
    private function __construct(
        public string $ip,
        public ?string $device,
        public ?string $deviceName,
        public ?string $appVersion,
        public ?string $appSignature,
        public int $premiumUses,
    ) {}

    public static function from(Request $request): self
    {
        $device = strtolower((string) $request->header('X-Device-Id'));

        return new self(
            ip: self::ip($request),
            device: preg_match('/^[a-f0-9]{64}$/', $device) === 1 ? $device : null,
            deviceName: self::text($request, 'X-Device-Name', 160),
            appVersion: self::text($request, 'X-App-Version', 20),
            appSignature: self::text($request, 'X-App-Signature', 64),
            premiumUses: min(1_000_000, max(0, (int) $request->header('X-Premium-Uses'))),
        );
    }

    /**
     * Cloudflare, in front of the host, sets this header itself, so callers can't fake it.
     */
    public static function ip(Request $request): string
    {
        $ip = $request->header('CF-Connecting-IP');

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : (string) $request->ip();
    }

    private static function text(Request $request, string $header, int $length): ?string
    {
        $text = trim((string) preg_replace('/[^\x20-\x7E]+/', '', (string) $request->header($header)));

        return $text === '' ? null : Str::limit($text, $length, '');
    }
}
