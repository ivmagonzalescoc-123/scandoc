<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActivityType;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Support\Visitor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

class LoginHistoryController extends Controller
{
    /**
     * What people see of their own account. Signs of cheating are left out:
     * those are for staff, and showing them would warn whoever cheats.
     */
    private const SHOWN = [
        ActivityType::Registered,
        ActivityType::Login,
        ActivityType::LoginFailed,
        ActivityType::PasswordGuessing,
        ActivityType::PasswordChanged,
    ];

    /**
     * Someone's own logins and wrong passwords, newest first, to notice when
     * another person tries to use the account.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $thisPhone = Visitor::from($request)->device;
        $phones = $user->devices()->get(['identifier', 'created_at']);

        $entries = $user->activities()->whereIn('type', self::SHOWN)->latest('id')->paginate(30)
            ->through(fn (Activity $entry) => [
                'id' => $entry->id,
                'type' => $entry->type->value,
                'unusual' => $entry->unusual,
                'ip' => $entry->ip,
                'device_name' => $entry->device_name,
                'this_phone' => $entry->device !== null && $entry->device === $thisPhone,
                'new_phone' => $entry->isOnNewPhone($phones),
                'created_at' => $entry->created_at->toIso8601String(),
            ]);

        return JsonResource::collection($entries);
    }
}
